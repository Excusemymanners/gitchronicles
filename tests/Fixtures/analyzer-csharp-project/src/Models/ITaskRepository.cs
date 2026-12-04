namespace TaskBoard.Models
{
    public interface ITaskRepository
    {
        TaskItem Find(int id);
        void Add(TaskItem item);
    }
}
